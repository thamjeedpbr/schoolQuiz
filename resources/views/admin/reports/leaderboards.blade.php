@extends('admin.layout')

@section('title', 'Leaderboards')
@section('heading', 'Leaderboards')
@section('subheading', 'Built from the daily rollup on a schedule, never computed live.')

@section('content')
    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <x-admin.field name="scope" label="Scope" type="select" required :options="$scopes" :value="$scope->value" />
        <x-admin.field name="period" label="Period" type="select" required :options="$periods" :value="$period->value" />
        <x-admin.field name="subject_id" label="Subject" type="select" :options="$subjectOptions" :value="request('subject_id')" placeholder="All subjects" />
        <x-admin.field name="exam_category_id" label="Exam" type="select" :options="$categoryOptions" :value="request('exam_category_id')" placeholder="All exams" />
        <div class="flex items-end gap-2">
            <button class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Show</button>
            <a href="{{ route('admin.reports.leaderboards') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    <p class="text-sm text-slate-500">
        {{ $scope->label() }} &middot; {{ $period->label() }} &middot; {{ $periodKey }}
        &middot; {{ number_format($entries->total()) }} placings
    </p>

    <div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 text-slate-600 text-left">
            <tr>
                <th class="px-4 py-2.5 font-medium">Rank</th>
                <th class="px-4 py-2.5 font-medium">Student</th>
                <th class="px-4 py-2.5 font-medium">Class</th>
                <th class="px-4 py-2.5 font-medium">School</th>
                <th class="px-4 py-2.5 font-medium text-right">Points</th>
                <th class="px-4 py-2.5 font-medium text-right">Answered</th>
                <th class="px-4 py-2.5 font-medium text-right">Accuracy</th>
            </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @forelse ($entries as $entry)
                <tr class="hover:bg-slate-50">
                    <td class="px-4 py-2.5 font-medium">{{ $entry->rank }}</td>
                    <td class="px-4 py-2.5">
                        <a href="{{ route('admin.users.show', $entry->student_id) }}" class="text-slate-800 hover:underline">
                            {{ $entry->student?->name }}
                        </a>
                    </td>
                    <td class="px-4 py-2.5">Class {{ $entry->student?->grade?->number }}</td>
                    <td class="px-4 py-2.5 min-w-48 whitespace-normal">{{ $entry->student?->school?->name_en ?? '—' }}</td>
                    <td class="px-4 py-2.5 text-right">{{ number_format($entry->points) }}</td>
                    <td class="px-4 py-2.5 text-right">{{ number_format($entry->answered) }}</td>
                    <td class="px-4 py-2.5 text-right">{{ $entry->accuracy }}%</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7" class="px-4 py-10 text-center text-slate-500">
                        No board here yet. Boards are built by
                        <code class="text-xs">php artisan quiz:rebuild-leaderboards</code>,
                        which runs on a schedule.
                    </td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @if ($entries->hasPages())<div class="mt-4">{{ $entries->links() }}</div>@endif
@endsection
