@extends('admin.layout')

@section('title', 'Subject report')
@section('heading', 'Subject report')
@section('subheading', "Activity between {$from} and {$to}.")

@section('content')
    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-4">
        <x-admin.field name="from" label="From" type="date" :value="$from" />
        <x-admin.field name="to" label="To" type="date" :value="$to" />
        <div class="flex items-end gap-2">
            <button class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Show</button>
            <a href="{{ route('admin.reports.subjects') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    <div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 text-slate-600 text-left">
            <tr>
                <th class="px-4 py-2.5 font-medium">Subject</th>
                <th class="px-4 py-2.5 font-medium text-right">Students</th>
                <th class="px-4 py-2.5 font-medium text-right">Answered</th>
                <th class="px-4 py-2.5 font-medium text-right">Correct</th>
                <th class="px-4 py-2.5 font-medium text-right">Accuracy</th>
                <th class="px-4 py-2.5 font-medium text-right">Points</th>
            </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @forelse ($rows as $row)
                <tr>
                    {{-- get(), not [$id]: stats outlive a deleted subject, and indexing a
                         Collection by a missing key throws rather than returning null. --}}
                    <td class="px-4 py-2.5">
                        {{ $subjects->get($row->subject_id)?->translate('name') ?? "Deleted subject (#{$row->subject_id})" }}
                    </td>
                    <td class="px-4 py-2.5 text-right">{{ number_format($row->students) }}</td>
                    <td class="px-4 py-2.5 text-right">{{ number_format($row->answered) }}</td>
                    <td class="px-4 py-2.5 text-right">{{ number_format($row->correct) }}</td>
                    <td class="px-4 py-2.5 text-right">
                        {{ $row->answered > 0 ? round($row->correct / $row->answered * 100, 1) : 0 }}%
                    </td>
                    <td class="px-4 py-2.5 text-right">{{ number_format($row->points) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="px-4 py-10 text-center text-slate-500">No activity in this range.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endsection
