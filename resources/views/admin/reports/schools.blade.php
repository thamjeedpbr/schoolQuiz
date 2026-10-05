@extends('admin.layout')

@section('title', 'School report')
@section('heading', 'Schools and districts')
@section('subheading', "Activity between {$from} and {$to}.")

@section('content')
    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-4">
        <x-admin.field name="from" label="From" type="date" :value="$from" />
        <x-admin.field name="to" label="To" type="date" :value="$to" />
        <div class="flex items-end gap-2">
            <button class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Show</button>
            <a href="{{ route('admin.reports.schools') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
            <div class="px-4 py-3 border-b border-slate-200"><h2 class="font-medium text-slate-900">Top schools</h2></div>
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-600 text-left">
                <tr>
                    <th class="px-4 py-2 font-medium">School</th>
                    <th class="px-4 py-2 font-medium text-right">Students</th>
                    <th class="px-4 py-2 font-medium text-right">Answered</th>
                    <th class="px-4 py-2 font-medium text-right">Points</th>
                </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($schools as $row)
                    <tr>
                        <td class="px-4 py-2 min-w-48 whitespace-normal">{{ $schoolNames[$row->school_id] ?? '—' }}</td>
                        <td class="px-4 py-2 text-right">{{ number_format($row->students) }}</td>
                        <td class="px-4 py-2 text-right">{{ number_format($row->answered) }}</td>
                        <td class="px-4 py-2 text-right">{{ number_format($row->points) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-8 text-center text-slate-500">No school activity yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        <div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
            <div class="px-4 py-3 border-b border-slate-200"><h2 class="font-medium text-slate-900">Districts</h2></div>
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-600 text-left">
                <tr>
                    <th class="px-4 py-2 font-medium">District</th>
                    <th class="px-4 py-2 font-medium text-right">Students</th>
                    <th class="px-4 py-2 font-medium text-right">Answered</th>
                    <th class="px-4 py-2 font-medium text-right">Points</th>
                </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($districts as $row)
                    <tr>
                        <td class="px-4 py-2">{{ $districtNames[$row->district_id] ?? '—' }}</td>
                        <td class="px-4 py-2 text-right">{{ number_format($row->students) }}</td>
                        <td class="px-4 py-2 text-right">{{ number_format($row->answered) }}</td>
                        <td class="px-4 py-2 text-right">{{ number_format($row->points) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-8 text-center text-slate-500">No district activity yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
