@extends('admin.layout')

@section('title', 'Students')
@section('heading', 'Students')
@section('subheading', 'Children on parent accounts. Look one up, see their activity, edit their profile, suspend them. Progress is derived from what they actually did and is not editable.')

@section('content')
    <form method="GET" data-filters class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
        <x-admin.field name="search" label="Name, email or phone" :value="request('search')" />
        <x-admin.field name="sort" label="Order" type="select" :options="['active' => 'Recently active']" :value="request('sort')" placeholder="Newest first" />
        <x-admin.field name="grade_id" label="Class" type="select" :options="$grades" :value="request('grade_id')" placeholder="Any class" />
        <x-admin.field name="district_id" label="District" type="select" :options="$districts" :value="request('district_id')" placeholder="Any district" />
        <x-admin.field name="status" label="Status" type="select" :options="$statuses" :value="request('status')" placeholder="Any status" />
        <div class="flex items-end gap-2">
            <button type="submit" class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Filter</button>
            <a href="{{ route('admin.users.index') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    <p class="text-sm text-slate-500">{{ number_format($users->total()) }} students</p>

    <div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-600 text-left">
                <tr>
                    <th class="px-4 py-2.5 font-medium">Name</th>
                    <th class="px-4 py-2.5 font-medium">App</th>
                    <th class="px-4 py-2.5 font-medium">Class</th>
                    <th class="px-4 py-2.5 font-medium">Exam</th>
                    <th class="px-4 py-2.5 font-medium">School</th>
                    <th class="px-4 py-2.5 font-medium text-right">Points</th>
                    <th class="px-4 py-2.5 font-medium text-right">Answered</th>
                    <th class="px-4 py-2.5 font-medium">Last active</th>
                    <th class="px-4 py-2.5 font-medium">Status</th>
                    <th class="px-4 py-2.5 font-medium text-right">Actions</th>
                </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($users as $student)
                    <tr class="hover:bg-slate-50">
                        <td class="px-4 py-2.5">
                            <a href="{{ route('admin.users.show', $student) }}" class="text-slate-800 hover:underline">
                                {{ $student->name }}
                            </a>
                            <p class="text-xs text-slate-500">{{ $student->account?->email ?? $student->account?->phone }}</p>
                        </td>
                        <td class="px-4 py-2.5">
                            <div class="flex gap-1">
                                @forelse ($student->appPlatforms() as $platform)
                                    <x-admin.device-icon :platform="$platform" />
                                @empty
                                    <span class="text-slate-400" title="Not signed in on a known app">—</span>
                                @endforelse
                            </div>
                        </td>
                        <td class="px-4 py-2.5">Class {{ $student->grade?->number }}</td>
                        <td class="px-4 py-2.5">{{ $student->examCategory?->code ?? '—' }}</td>
                        <td class="px-4 py-2.5 min-w-48 whitespace-normal">{{ $student->schoolLabel() ?? '—' }}</td>
                        <td class="px-4 py-2.5 text-right">{{ number_format($student->points_total) }}</td>
                        <td class="px-4 py-2.5 text-right">{{ number_format($student->total_answered) }}</td>
                        @php
                            // Answering or signing in - whichever was later.
                            $seen = collect([$student->last_active_at, $student->account?->last_active_at])->filter()->max();
                        @endphp
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            @if ($seen)
                                <span title="{{ $seen->format('d M Y, h:i A') }}">{{ $seen->diffForHumans() }}</span>
                            @else
                                <span class="text-slate-400">Never</span>
                            @endif
                        </td>
                        <td class="px-4 py-2.5">
                            <span class="rounded px-2 py-0.5 text-xs font-medium {{ $student->status->value === 'active' ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-700' }}">
                                {{ $student->status->label() }}
                            </span>
                        </td>
                        <td class="px-4 py-2.5 text-right">
                            <a href="{{ route('admin.users.show', $student) }}"
                               class="text-slate-700 hover:text-slate-900 underline">View</a>
                            @can('manage-records', App\Models\Student::class)
                                <a href="{{ route('admin.users.edit', $student) }}"
                                   class="ml-2 text-slate-700 hover:text-slate-900 underline">Edit</a>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="10" class="px-4 py-10 text-center text-slate-500">No students match those filters.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($users->hasPages())
        <div class="mt-4">{{ $users->links() }}</div>
    @endif
@endsection
