@extends('admin.layout')

@section('title', $student->name)
@section('heading', $student->name)
@section('subheading', 'Class '.$student->grade?->number.' · '.($student->examCategory?->code ?? 'no exam category').' · '.($student->schoolLabel() ?? 'no school'))

@section('actions')
    <a href="{{ route('admin.users.index') }}" class="text-sm text-slate-600 underline">Back to students</a>
@endsection

@section('content')
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ([
            'Points' => $student->profile?->points_total ?? 0,
            'XP' => $student->profile?->xp_total ?? 0,
            'Level' => $student->profile?->level ?? 1,
            'Day streak' => $student->profile?->streak_current ?? 0,
            'Answered' => $student->profile?->total_answered ?? 0,
            'Correct' => $student->profile?->total_correct ?? 0,
            'Wrong' => $student->profile?->total_wrong ?? 0,
            'Accuracy %' => $student->profile?->accuracy ?? 0,
        ] as $label => $value)
            <div class="bg-white border border-slate-200 rounded shadow-sm p-4">
                <p class="text-sm text-slate-500">{{ $label }}</p>
                <p class="mt-1 text-xl font-semibold text-slate-900">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="bg-white border border-slate-200 rounded shadow-sm">
            <div class="px-4 py-3 border-b border-slate-200">
                <h2 class="font-medium text-slate-900">Subjects</h2>
                <p class="text-xs text-slate-500">The band a student sits in decides which questions they are served next.</p>
            </div>
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-600 text-left">
                <tr>
                    <th class="px-4 py-2 font-medium">Subject</th>
                    <th class="px-4 py-2 font-medium">Band</th>
                    <th class="px-4 py-2 font-medium text-right">Answered</th>
                    <th class="px-4 py-2 font-medium text-right">Accuracy</th>
                </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($subjects as $progress)
                    <tr>
                        <td class="px-4 py-2">{{ $progress->subject?->translate('name') }}</td>
                        <td class="px-4 py-2">{{ $progress->current_difficulty->label() }}</td>
                        <td class="px-4 py-2 text-right">{{ $progress->answered }}</td>
                        <td class="px-4 py-2 text-right">{{ $progress->accuracy }}%</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-8 text-center text-slate-500">No activity yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        <div class="bg-white border border-slate-200 rounded shadow-sm">
            <div class="px-4 py-3 border-b border-slate-200">
                <h2 class="font-medium text-slate-900">Recent answers</h2>
            </div>
            <ul class="divide-y divide-slate-100 text-sm max-h-96 overflow-y-auto">
                @forelse ($recent as $response)
                    <li class="px-4 py-2 flex items-start gap-3">
                        <span class="mt-0.5 shrink-0 rounded px-1.5 py-0.5 text-xs font-medium {{ $response->is_correct ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' }}">
                            {{ $response->is_correct ? 'right' : 'wrong' }}
                        </span>
                        <div class="min-w-0">
                            <p class="text-slate-800">{{ \Illuminate\Support\Str::limit($response->question?->body, 70) }}</p>
                            <p class="text-xs text-slate-500">
                                attempt {{ $response->attempt_number }} &middot;
                                {{ $response->points_awarded }} pts &middot;
                                {{ $response->answered_at?->diffForHumans() }}
                            </p>
                        </div>
                    </li>
                @empty
                    <li class="px-4 py-8 text-center text-slate-500">No answers yet.</li>
                @endforelse
            </ul>
        </div>
    </div>

    <div class="bg-white border border-slate-200 rounded shadow-sm p-5 max-w-md">
        <h2 class="font-medium text-slate-900">Account status</h2>
        <p class="text-xs text-slate-500 mb-3">A suspended student cannot sign in. Their answers and history are kept.</p>

        <form method="POST" action="{{ route('admin.users.status', $student) }}" class="flex items-end gap-2">
            @csrf
            @method('PATCH')
            <div class="flex-1">
                <x-admin.field name="status" label="Status" type="select" required
                               :options="$statuses" :value="$student->status->value" />
            </div>
            <button class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Save</button>
        </form>
    </div>
@endsection
