@extends('admin.layout')

@section('title', 'Question bank counts')
@section('heading', 'Question bank counts')
@section('subheading', 'How many questions there are, by level, subject, class and every other tag. Pick something to narrow every count below.')

@use('App\Services\Reports\QuestionBankCounts')
@use('Illuminate\Support\Arr')

@php
    // This page, with one filter added or taken away.
    $drill = fn (string $dimension, string $value): string => route('admin.reports.question-bank', [...$filters, $dimension => $value]);
    $without = fn (string $dimension): string => route('admin.reports.question-bank', Arr::except($filters, $dimension));

    // The question list showing exactly the questions a number counts. Archived
    // ones are left out here unless a status is picked, so the list is told the same.
    $list = function (array $extra = [], bool $live = false) use ($filters): string {
        $query = [...$filters, ...$extra];
        $query['status'] ??= 'current';

        if ($live) {
            $query['status'] = 'active';
            $query['verified'] = 'yes';
        }

        return route('admin.questions.index', $query);
    };

    $n = fn (int $value): string => number_format($value);
@endphp

@section('content')
    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        @foreach (QuestionBankCounts::DIMENSIONS as $dimension => $label)
            <x-admin.field :name="$dimension" :label="$label" type="select" :options="$options[$dimension]"
                           :value="$filters[$dimension] ?? null"
                           :placeholder="$dimension === 'status' ? 'Any status but archived' : 'All'" />
        @endforeach
        <div class="flex items-end gap-2 sm:col-span-2 lg:col-span-4">
            <button class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Show counts</button>
            <a href="{{ route('admin.reports.question-bank') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    {{-- What is picked, readable at a glance, each removable on its own. --}}
    <div class="flex flex-wrap items-center gap-2 text-sm">
        <span class="text-slate-500">Counting:</span>
        @forelse ($filters as $dimension => $value)
            <a href="{{ $without($dimension) }}" title="Remove this filter"
               class="inline-flex items-center gap-1.5 rounded-full border border-slate-300 bg-white px-3 py-1 text-slate-700 hover:border-rose-300 hover:text-rose-700">
                <span class="text-slate-400">{{ QuestionBankCounts::DIMENSIONS[$dimension] }}:</span>
                {{ $counts->label($dimension, $value) }}
                <span aria-hidden="true">×</span>
            </a>
        @empty
            <span class="font-medium text-slate-700">the whole bank</span>
            <span class="text-slate-400">(archived questions left out)</span>
        @endforelse
    </div>

    {{-- The headline numbers. --}}
    <div class="grid gap-3 grid-cols-2 md:grid-cols-3 xl:grid-cols-6">
        @php
            $cards = [
                ['Total questions', $summary['total'], $list(), 'text-slate-900', 'Everything in this selection'],
                ['Live', $summary['live'], $list(live: true), 'text-emerald-700', 'Published and verified - students get these'],
                ['Not verified', $summary['unverified'], $list(['verified' => 'no']), 'text-amber-700', 'Waiting for someone to check the answer key'],
                ['Draft', $summary['draft'], $list(['status' => 'draft']), 'text-slate-700', 'Not published yet'],
                ['Inactive', $summary['inactive'], $list(['status' => 'inactive']), 'text-slate-700', 'Unpublished'],
                ['Archived', $summary['archived'], $list(['status' => 'archived']), 'text-slate-400', 'Retired - not in the total'],
            ];
        @endphp
        @foreach ($cards as [$label, $value, $url, $colour, $help])
            <a href="{{ $url }}" class="block rounded border border-slate-200 bg-white p-4 shadow-sm hover:border-slate-400">
                <div class="text-xs font-medium uppercase tracking-wide text-slate-500">{{ $label }}</div>
                <div class="mt-1 text-2xl font-semibold {{ $colour }}">{{ $n($value) }}</div>
                <div class="mt-1 text-xs text-slate-400">{{ $help }}</div>
            </a>
        @endforeach
    </div>

    {{-- Subject x class: the one view that answers "where is the bank thin?" --}}
    <div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
        <div class="flex flex-wrap items-baseline justify-between gap-2 px-4 py-3 border-b border-slate-100">
            <h2 class="font-semibold text-slate-800">Subject × class</h2>
            <p class="text-xs text-slate-500">Big number = total, small green number = live. Empty cells are gaps in the bank.</p>
        </div>
        @if ($matrix['rows'] === [])
            <p class="px-4 py-10 text-center text-sm text-slate-500">No questions match this selection.</p>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                    <tr>
                        <th class="sticky left-0 bg-slate-50 px-4 py-2.5 text-left font-medium">Subject</th>
                        @foreach ($matrix['columns'] as $column)
                            <th class="px-3 py-2.5 text-right font-medium whitespace-nowrap">
                                <a href="{{ $drill('grade_id', $column['value']) }}" class="hover:underline">
                                    {{ $column['value'] === QuestionBankCounts::NONE ? 'Any class' : $column['label'] }}
                                </a>
                            </th>
                        @endforeach
                        <th class="px-4 py-2.5 text-right font-semibold text-slate-800">Total</th>
                    </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                    @foreach ($matrix['rows'] as $row)
                        <tr class="hover:bg-slate-50">
                            <td class="sticky left-0 bg-white px-4 py-2 font-medium text-slate-700 whitespace-nowrap">
                                <a href="{{ $drill('subject_id', $row['value']) }}" class="hover:underline">{{ $row['label'] }}</a>
                            </td>
                            @foreach ($matrix['columns'] as $column)
                                @php $cell = $matrix['cells'][$row['value']][$column['value']] ?? null; @endphp
                                <td class="px-3 py-2 text-right tabular-nums {{ $cell ? '' : 'bg-rose-50/60' }}">
                                    @if ($cell)
                                        <a href="{{ $list(['subject_id' => $row['value'], 'grade_id' => $column['value']]) }}"
                                           class="text-slate-800 hover:underline">{{ $n($cell['total']) }}</a>
                                        <div class="text-xs text-emerald-600">{{ $n($cell['live']) }}</div>
                                    @else
                                        <span class="text-slate-300">–</span>
                                    @endif
                                </td>
                            @endforeach
                            <td class="px-4 py-2 text-right tabular-nums font-semibold">
                                {{ $n($matrix['rowTotals'][$row['value']]['total']) }}
                                <div class="text-xs font-normal text-emerald-600">{{ $n($matrix['rowTotals'][$row['value']]['live']) }}</div>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                    <tfoot class="bg-slate-50 font-semibold">
                    <tr>
                        <td class="sticky left-0 bg-slate-50 px-4 py-2.5">Total</td>
                        @foreach ($matrix['columns'] as $column)
                            <td class="px-3 py-2.5 text-right tabular-nums">
                                {{ $n($matrix['columnTotals'][$column['value']]['total']) }}
                                <div class="text-xs font-normal text-emerald-600">{{ $n($matrix['columnTotals'][$column['value']]['live']) }}</div>
                            </td>
                        @endforeach
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ $n($summary['total']) }}
                            <div class="text-xs font-normal text-emerald-600">{{ $n($summary['live']) }}</div>
                        </td>
                    </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </div>

    {{-- One table per tag. Click a name to narrow the whole page to it; click a
         number to open those questions. --}}
    <p class="text-sm text-slate-500">
        Click a <strong>name</strong> to narrow every count to it - e.g. a level, then a subject inside it.
        Click a <strong>number</strong> to open those questions. Each table ignores its own filter, so you can always switch.
    </p>

    <div class="grid gap-4 lg:grid-cols-2">
        @foreach ($breakdowns as $dimension => $breakdown)
            @php $max = max([1, ...array_column($breakdown['rows'], 'total')]); @endphp
            <div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
                <div class="flex items-baseline justify-between px-4 py-3 border-b border-slate-100">
                    <h2 class="font-semibold text-slate-800">{{ $breakdown['label'] }}</h2>
                    @isset($filters[$dimension])
                        <a href="{{ $without($dimension) }}" class="text-xs text-slate-500 underline">Show all</a>
                    @endisset
                </div>
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-slate-600 text-left">
                    <tr>
                        <th class="px-4 py-2 font-medium">{{ $breakdown['label'] }}</th>
                        <th class="px-4 py-2 font-medium text-right w-24">Total</th>
                        <th class="px-4 py-2 font-medium text-right w-24">Live</th>
                    </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                    @forelse ($breakdown['rows'] as $row)
                        <tr class="{{ $row['selected'] ? 'bg-sky-50' : 'hover:bg-slate-50' }}">
                            <td class="px-4 py-2">
                                <a href="{{ $row['selected'] ? $without($dimension) : $drill($dimension, $row['value']) }}"
                                   class="{{ $row['selected'] ? 'font-semibold text-sky-800' : 'text-slate-700' }} hover:underline">
                                    {{ $row['label'] }}
                                </a>
                                {{-- Share of this table, so the thin spots stand out. --}}
                                <div class="mt-1 h-1.5 rounded-full bg-slate-100">
                                    <div class="h-1.5 rounded-full bg-slate-400" style="width: {{ round($row['total'] / $max * 100, 1) }}%"></div>
                                </div>
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                <a href="{{ $list([$dimension => $row['value']]) }}" class="text-slate-800 hover:underline">{{ $n($row['total']) }}</a>
                            </td>
                            <td class="px-4 py-2 text-right tabular-nums">
                                <a href="{{ $list([$dimension => $row['value']], live: true) }}"
                                   class="{{ $row['live'] === 0 ? 'text-rose-600' : 'text-emerald-700' }} hover:underline">{{ $n($row['live']) }}</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="px-4 py-6 text-center text-slate-500">No questions match.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        @endforeach
    </div>
@endsection
