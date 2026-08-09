@extends('admin.layout')

@section('title', 'Questions')
@section('heading', 'Question bank')
@section('subheading', 'A question is written in one medium. Malayalam and English versions are separate records.')

@section('actions')
    {{-- The three ways into the bank sit together: by hand, by spreadsheet, by
         AI. They used to be split between this bar and the sidebar, which read
         as though the panel had more than one question bank. --}}
    <a href="{{ route('admin.ai.generate') }}"
       class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
        Generate with AI
    </a>
    <a href="{{ route('admin.questions.import.form') }}"
       class="rounded border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
        Import from Excel
    </a>
    <a href="{{ route('admin.questions.create') }}"
       class="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700">
        Add question
    </a>
@endsection

@section('content')
    <form method="GET" class="bg-white border border-slate-200 rounded shadow-sm p-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <x-admin.field name="search" label="Search text" :value="request('search')" />
        <x-admin.field name="medium" label="Medium" type="select" :options="$mediums" :value="request('medium')" placeholder="Any medium" />
        <x-admin.field name="status" label="Status" type="select" :options="$statuses" :value="request('status')" placeholder="Any status" />
        {{-- "none" finds the class-less ones, which is otherwise impossible: an
             empty filter means "do not filter", not "has no class". --}}
        <x-admin.field name="grade_id" label="Class" type="select"
                       :options="['none' => 'No class (everyone)'] + $grades"
                       :value="request('grade_id')" placeholder="Any class" />
        <x-admin.field name="subject_id" label="Subject" type="select" :options="$subjects" :value="request('subject_id')" placeholder="Any subject" />
        <x-admin.field name="type" label="Type" type="select" :options="$types" :value="request('type')" placeholder="Any type" />
        <x-admin.field name="difficulty" label="Difficulty" type="select" :options="$difficulties" :value="request('difficulty')" placeholder="Any difficulty" />
        <x-admin.field name="level_id" label="XP level" type="select" :options="$levels" :value="request('level_id')" placeholder="Any level" />

        <div class="flex items-end gap-2">
            <button type="submit" class="rounded bg-slate-800 px-4 py-2 text-sm text-white hover:bg-slate-700">Filter</button>
            <a href="{{ route('admin.questions.index') }}" class="text-sm text-slate-600 underline">Reset</a>
        </div>
    </form>

    <p class="text-sm text-slate-500">{{ number_format($questions->total()) }} questions</p>

    <div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 text-slate-600 text-left">
                <tr>
                    <th class="px-4 py-2.5 font-medium">Question</th>
                    <th class="px-4 py-2.5 font-medium">Class / Subject</th>
                    <th class="px-4 py-2.5 font-medium">Type</th>
                    <th class="px-4 py-2.5 font-medium">Medium</th>
                    <th class="px-4 py-2.5 font-medium">Status</th>
                    <th class="px-4 py-2.5 font-medium text-right">Actions</th>
                </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                @forelse ($questions as $question)
                    <tr class="hover:bg-slate-50">
                        <td class="px-4 py-2.5 max-w-md">
                            <a href="{{ route('admin.questions.edit', $question) }}" class="text-slate-800 hover:underline">
                                {{ \Illuminate\Support\Str::limit($question->body, 80) }}
                            </a>
                            @if ($question->translation_group_id)
                                <span class="ml-1 text-xs text-slate-400">linked</span>
                            @endif
                        </td>
                        <td class="px-4 py-2.5 whitespace-nowrap text-slate-600">
                            {{-- A question with no class is served to every student,
                                 so the list says that rather than "Class " with a
                                 blank where a number should be. --}}
                            @if ($question->grade)
                                Class {{ $question->grade->number }}
                            @else
                                <span class="font-medium text-indigo-700">Any class</span>
                            @endif
                            <br>
                            <span class="text-xs">{{ $question->subject?->translate('name') }}</span>
                        </td>
                        <td class="px-4 py-2.5 whitespace-nowrap text-slate-600">
                            {{ $question->type->label() }}<br>
                            <span class="text-xs">{{ $question->difficulty->label() }}</span>
                        </td>
                        <td class="px-4 py-2.5 uppercase text-slate-600">{{ $question->medium->value }}</td>
                        <td class="px-4 py-2.5">
                            @php
                                $tone = match ($question->status->value) {
                                    'active' => 'bg-emerald-100 text-emerald-800',
                                    'draft' => 'bg-amber-100 text-amber-800',
                                    default => 'bg-slate-200 text-slate-700',
                                };
                            @endphp
                            <span class="rounded px-2 py-0.5 text-xs font-medium {{ $tone }}">
                                {{ $question->status->label() }}
                            </span>
                        </td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap">
                            @if ($question->status->value !== 'active')
                                <form method="POST" action="{{ route('admin.questions.activate', $question) }}" class="inline">
                                    @csrf
                                    <button class="text-emerald-700 hover:text-emerald-900 underline">Publish</button>
                                </form>
                            @else
                                <form method="POST" action="{{ route('admin.questions.deactivate', $question) }}" class="inline">
                                    @csrf
                                    <button class="text-amber-700 hover:text-amber-900 underline">Unpublish</button>
                                </form>
                            @endif
                            <a href="{{ route('admin.questions.edit', $question) }}"
                               class="ml-2 text-slate-700 hover:text-slate-900 underline">Edit</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-10 text-center text-slate-500">No questions match those filters.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($questions->hasPages())
        <div class="mt-4">{{ $questions->links() }}</div>
    @endif
@endsection
